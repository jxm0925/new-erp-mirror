<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // DDL 在 MySQL 独立提交。先确认退役名录可读，重入时只补缺列，后续回填一起提交。
        $regions = json_decode(file_get_contents(database_path('seeders/data/erp_regions_retired.json')), true, flags: JSON_THROW_ON_ERROR);
        $retired = array_column($regions, 'id');
        if (!$retired || count($retired) !== count($regions)) {
            throw new RuntimeException('退役地区名录不完整。');
        }
        if (!Schema::hasColumn('erp_departments', 'trade_type')) {
            Schema::table('erp_departments', fn (Blueprint $t) => $t->string('trade_type', 30)->nullable()->after('status'));
        }
        if (!Schema::hasColumn('erp_crm_customer_pools', 'default_scopes')) {
            Schema::table('erp_crm_customer_pools', fn (Blueprint $t) => $t->json('default_scopes')->nullable()->after('applicable_scopes'));
        }
        $existing = Schema::getColumnListing('erp_regions');
        Schema::table('erp_regions', function (Blueprint $t) use ($existing) {
            if (!in_array('iso_code', $existing, true)) $t->string('iso_code', 16)->nullable()->after('level');
            $after = 'iso_code';
            foreach (['is_default', 'require_leaf_address', 'is_retired'] as $column) {
                if (!in_array($column, $existing, true)) $t->boolean($column)->default(false)->after($after);
                $after = $column;
            }
        });
        if (!Schema::hasColumn('erp_product_order_configs', 'custom_options_json')) {
            Schema::table('erp_product_order_configs', fn (Blueprint $t) => $t->json('custom_options_json')->nullable()->after('need_pump_mode'));
        }
        if (DB::connection()->pretending() || Schema::getColumnType('erp_aftersales_actions', 'compensation_method', true) === 'varchar(20)') {
            Schema::table('erp_aftersales_actions', fn (Blueprint $t) => $t->string('compensation_method', 60)->nullable()->change());
        }
        if (DB::connection()->pretending()) return;

        DB::transaction(function () use ($retired) {
            foreach (['外贸' => [35, 36, 37, 38], '内贸业务' => [39], '内贸销售' => [31]] as $type => $ids) {
                DB::table('erp_departments')->whereIn('legacy_id', $ids)->whereNull('trade_type')->update(['trade_type' => $type]);
            }
            foreach (['NEW_FAST_4H' => 'lead', 'PUSH_48H' => 'opportunity', 'DELIVERY_TRACK' => 'customer'] as $code => $scope) {
                DB::table('erp_crm_customer_pools')->where('pool_code', $code)->where('status', 'enabled')
                    ->whereJsonContains('applicable_scopes', $scope)->whereNull('default_scopes')
                    ->update(['default_scopes' => json_encode([$scope], JSON_THROW_ON_ERROR)]);
            }
            DB::table('erp_regions')->where('id', 8)->whereNull('iso_code')
                ->update(['iso_code' => 'CN', 'is_default' => 1, 'require_leaf_address' => 1]);
            DB::table('erp_regions')->whereIn('id', $retired)->where('is_retired', 0)->update(['is_retired' => 1]);

            foreach ($this->defaults() as $group => $settings) {
                foreach ($settings as $key => [$description, $value]) {
                    $id = ['setting_group' => $group, 'setting_key' => $key];
                    if (DB::table('erp_system_settings')->where($id)->lockForUpdate()->exists()) continue;
                    DB::table('erp_system_settings')->insert($id + [
                        'description' => $description, 'business_version' => 1,
                        'setting_value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    private function defaults(): array
    {
        // CRM 历史表和工具都直接保存中文值。售后则保存编码，中文展示名与编码分开维护。
        $options = static function (array $labels): array {
            $rows = [];
            foreach ($labels as $code => $label) {
                $rows[] = ['code' => $code, 'label' => $label, 'enabled' => true, 'is_system' => true, 'sort_order' => (count($rows) + 1) * 10];
            }
            return $rows;
        };
        return [
            'crm_rules' => [
                'lead_overdue_hours' => ['线索超期小时数', 4],
                'cockpit_rest_weekdays' => ['驾驶舱休息日', [0]],
                'cockpit_action_slots' => ['重点动作优先级', ['P1', 'P2', 'P3']],
                'customer_grades' => ['客户等级', ['A级', 'B级', 'C级', 'D级']],
                'customer_industries' => ['客户行业', ['水质处理', '连锁洗衣', '外贸出口', '企业自用', '政府单位', '农牧养殖', '商贸公司', '建筑施工', '加工配套', '未知']],
                'purchasing_powers' => ['采购力', ['P0 未知', 'P1 0-5万', 'P2 5-20万', 'P3 20-50万', 'P4 50万以上']],
                'followup_actions' => ['跟进动作', ['微信', '电话', '视频沟通', '上门/到店', '报价', '出方案', '发案例/证明', '样品/试用', '邀约参观', '售后回访', '内部协同', '其他']],
                'followup_blockers' => ['跟进卡点', ['无明显卡点', '客户未回复', '需求不清', '关键人未接触', '预算/价格', '产品/方案匹配', '安装/技术条件', '交期/库存', '竞品对比', '不愿交定金', '其他']],
                'industry_terms' => ['扩展行业词', ['products' => [], 'scenes' => [], 'public_terms' => []]],
            ],
            'sales_rules' => [
                'order_priorities' => ['订单优先级', [
                    ['level' => 1, 'label' => '特急', 'description' => '最优先安排生产', 'tag_type' => 'danger'],
                    ['level' => 2, 'label' => '加急', 'description' => '优先安排生产', 'tag_type' => 'warning'],
                    ['level' => 3, 'label' => '普通', 'description' => '按正常顺序安排', 'tag_type' => 'success'],
                    ['level' => 4, 'label' => '可延后', 'description' => '可延后安排生产', 'tag_type' => 'info'],
                ]],
                'order_attachment_policy' => ['销售附件规则', ['max_size_mb' => 50, 'allowed_extensions' => [
                    'jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
                    'txt', 'zip', 'rar', 'dwg', 'dxf', 'step', 'stp', 'igs', 'iges',
                ]]],
                'return_reasons' => ['退货原因', [
                    'sales' => ['商品质量问题', '客户多发', '包装破损', '发错商品', '客户拒收', '其他'],
                    'purchase' => ['质量问题', '采购错误', '规格不符', '包装破损', '供应商责任', '其他'],
                ]],
            ],
            'aftersales_rules' => [
                'issue_types' => ['问题类型', $options(['quality' => '质量故障', 'transport_damage' => '运输破损', 'wrong_shipment' => '错发漏发', 'installation' => '安装问题', 'consultation' => '使用咨询', 'other' => '其他'])],
                'warranty_statuses' => ['质保状态', $options(['in_warranty' => '保内', 'out_of_warranty' => '保外', 'pending_inspection' => '待检测'])],
                'responsibilities' => ['责任归属', $options(['factory_quality' => '工厂质量', 'carrier' => '物流公司', 'customer' => '客户原因', 'wrong_shipment' => '错发漏发', 'none' => '无责任'])],
                'return_methods' => ['退回方式', $options(['customer_ship' => '客户寄回', 'pickup' => '上门取回', 'with_reship' => '随补发带回'])],
                'freight_payers' => ['运费承担', $options(['company' => '公司承担', 'customer' => '客户承担', 'carrier' => '承运商承担'])],
                'package_methods' => ['包装方式', $options(['wooden_box' => '木箱', 'carton' => '纸箱', 'bare' => '裸装', 'other' => '其他'])],
                'attachment_policy' => ['售后附件规则', ['max_size_mb' => 50, 'allowed_extensions' => [
                    'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'mp4', 'mov', 'avi', 'webm', 'mpg', 'mpeg', 'wmv', 'mkv',
                    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt',
                ]]],
            ],
        ];
    }

    public function down(): void
    {
        throw new RuntimeException('业务归属、默认池与规则已用于业务追溯，禁止自动回退或截短补偿方式。');
    }
};
