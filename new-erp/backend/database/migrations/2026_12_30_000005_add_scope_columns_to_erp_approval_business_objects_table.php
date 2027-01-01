<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'erp_approval_business_objects';

    public function up(): void
    {
        // MySQL DDL 会隐式提交，允许从任一已完成列恢复，不回填或覆盖既有对象。
        foreach ([
            ['owner_column', 64, 'view_permission_code'],
            ['owner_column_type', 32, 'owner_column'],
            ['department_column', 64, 'owner_column_type'],
        ] as [$name, $length, $after]) {
            if (Schema::hasColumn(self::TABLE, $name)) continue;
            Schema::table(self::TABLE, function (Blueprint $table) use ($name, $length, $after) {
                $table->string($name, $length)->nullable()->after($after);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('审批归属配置已参与授权和派单，禁止自动删除。');
    }
};
