<?php

declare(strict_types=1);

// 系统岗位编码是下游选人与历史档案的关联键。展示信息只在初始化时用作默认值。
return [
    'types' => [
        [
            'code' => 'sales', 'name' => '销售员', 'icon' => 'el-icon-s-custom', 'sort_order' => 10,
            'description' => '负责客户跟进与销售订单。', 'is_system' => true, 'enabled' => true,
        ],
        [
            'code' => 'production_manager', 'name' => '生产负责人', 'icon' => 'el-icon-s-management', 'sort_order' => 20,
            'description' => '负责生产工单与生产安排。', 'is_system' => true, 'enabled' => true,
        ],
        [
            'code' => 'production_worker', 'name' => '生产工人', 'icon' => 'el-icon-s-tools', 'sort_order' => 30,
            'description' => '执行工序与协同作业。', 'is_system' => true, 'enabled' => true,
        ],
        [
            'code' => 'warehouse', 'name' => '仓管员', 'icon' => 'el-icon-box', 'sort_order' => 40,
            'description' => '负责仓库管理。', 'is_system' => true, 'enabled' => true,
        ],
        [
            'code' => 'purchase', 'name' => '采购员', 'icon' => 'el-icon-shopping-cart-2', 'sort_order' => 50,
            'description' => '负责采购业务。', 'is_system' => true, 'enabled' => true,
        ],
        [
            'code' => 'quality', 'name' => '质检员', 'icon' => 'el-icon-finished', 'sort_order' => 60,
            'description' => '负责质量检验。', 'is_system' => true, 'enabled' => true,
        ],
    ],
];
