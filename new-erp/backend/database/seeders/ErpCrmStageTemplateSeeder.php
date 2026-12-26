<?php

namespace Database\Seeders;

use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ErpCrmStageTemplateSeeder extends Seeder
{
    use RunsSafeSeed;

    private const DEPARTMENT_FALLBACKS = ['内贸销售C端' => 31, '内贸销售B端' => 39];

    /** 四类 CRM 初始配置共用。优先按现名匹配，改名后仅可回退到仍有效的原部门。 */
    public static function departmentScope(string $name, array $bound = []): ?string
    {
        $active = DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')
            ->where('legacy_id', '>', 0);
        $id = (clone $active)->where('name', $name)->orderBy('legacy_id')->value('legacy_id');
        if ($id === null && isset(self::DEPARTMENT_FALLBACKS[$name])) {
            $id = $active->where('legacy_id', self::DEPARTMENT_FALLBACKS[$name])->value('legacy_id');
        }

        // 已有启用模板的部门不能再绑定第二套模板。公司级统一存 SQL NULL。
        if ($id === null || in_array((int) $id, $bound, true)) {
            return null;
        }

        return json_encode([(int) $id], JSON_THROW_ON_ERROR);
    }

    private function seed(): void
    {
        $templates = [
            ['C_NINE_STEP', '内贸C端·销售九步法', '内贸销售C端', true, [
                ['step_1_self', '第1步｜营销自己', 'lead', '10%｜刚建立联系', 'contacted'],
                ['step_2_discover', '第2步｜发现需求', 'lead', '30%｜需求初步明确', 'contacted'],
                ['step_3_confirm', '第3步｜确认需求', 'lead', '50%｜方案匹配中', 'confirmed'],
                ['step_4_solution', '第4步｜产品方案', 'opportunity', '50%｜方案匹配中', 'proposal'],
                ['step_5_value', '第5步｜营销产品', 'opportunity', '65%｜认可方案', 'proposal'],
                ['step_6_consensus', '第6步｜达成共识', 'opportunity', '80%｜达成共识', 'negotiation'],
                ['step_7_commitment', '第7步｜要求承诺', 'opportunity', '90%｜承诺打款', 'negotiation'],
                ['step_8_closing', '第8步｜确认成交', 'opportunity', '100%｜确认成交', 'won'],
                ['step_9_advocacy', '第9步｜赢销企业', 'customer', '100%｜已成交', 'won'],
            ]],
            ['B_EIGHT_STEP', '内贸B端·8步推进', '内贸销售B端', false, [
                ['b_pending_contact', '待接触', 'lead', '0%｜待接触', 'recorded'],
                ['b_initial_contact', '初步联系', 'lead', '10%｜初步联系', 'contacted'],
                ['b_need_confirm', '需求确认', 'lead', '30%｜需求确认', 'confirmed'],
                ['b_solution_design', '方案设计', 'opportunity', '40%｜方案设计中', 'proposal'],
                ['b_solution_confirm', '方案确认', 'opportunity', '60%｜方案已确认', 'proposal'],
                ['b_price_confirm', '价格确认', 'opportunity', '75%｜价格确认中', 'negotiation'],
                ['b_contract_confirm', '合同确认', 'opportunity', '90%｜合同确认中', 'negotiation'],
                ['b_closed_won', '已成交', 'opportunity', '100%｜已成交', 'won'],
            ]],
        ];
        // 只补缺失档案；人工改名、停用、默认项与部门绑定均不能被初始化覆盖。
        $existing = DB::table('erp_crm_stage_templates')->orderBy('id')->lockForUpdate()->get();
        foreach ($templates as $index => [$code, $name, $departmentName, $isDefault, $stages]) {
            if ($existing->contains(fn ($row) => $row->code === $code || $row->name === $name)) {
                continue;
            }
            $bound = $existing->where('status', 'enabled')->flatMap(fn ($row) => json_decode($row->department_legacy_ids ?? '[]', true) ?: [])->map(fn ($id) => (int) $id)->all();
            $id = DB::table('erp_crm_stage_templates')->insertGetId([
                'code' => $code, 'name' => $name, 'department_legacy_ids' => self::departmentScope($departmentName, $bound),
                'is_default' => $isDefault && ! $existing->contains(fn ($row) => $row->status === 'enabled' && (bool) $row->is_default),
                'stages' => json_encode(array_map(fn ($stage, $position) => array_combine(['key', 'label', 'scope', 'probability', 'milestone'], $stage) + ['sort_order' => ($position + 1) * 10], $stages, array_keys($stages)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'enabled', 'sort_order' => ($index + 1) * 10, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $existing->push(DB::table('erp_crm_stage_templates')->find($id));
        }
    }
}
