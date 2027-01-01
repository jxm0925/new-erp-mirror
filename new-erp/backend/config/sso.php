<?php

$legacyAdminGroup = 'Admin group';

return [
    // No built-in secret: every environment must explicitly share its own key
    // with the trusted legacy ERP ticket issuer.
    'shared_secret' => env('SSO_SHARED_SECRET', ''),
    // 独立保留已迁入管理员的历史身份，修改映射不能撤掉原登录保障。
    'legacy_admin_group' => $legacyAdminGroup,
    'role_mapping' => [
        'rules' => [
            ['group_name' => $legacyAdminGroup, 'match' => 'exact', 'role_code' => 'admin'],
            ['group_name' => '销售负责人', 'match' => 'contains', 'role_code' => 'sales_manager'],
            ['group_name' => 'sales manager', 'match' => 'contains', 'role_code' => 'sales_manager'],
        ],
        'principal_role' => 'department_principal',
        'sales_role' => 'sales_user',
        'default_role' => 'production_operator',
    ],
    'ticket_ttl' => (int) env('SSO_TICKET_TTL', 300),
];
